# Milepost agent — Authenticode signing (Phase 1C readiness)

The manual signing workflow builds Agent 1.29.1, MSI 1.29.1.0 and Westy Companion 0.1.22 as one x64 package. Run `./agent/build-templates.ps1` from a clean release checkout. It writes `agent-template-core.msi`, a versioned byte-for-byte copy, and the `milepost.windows-packages.v2` catalog under `agent/dist/packages/<source commit>/`. The catalog archive holds the MSI in its `core/` subdirectory.

The MSI contains the service, RustDesk 1.4.8, Companion, its WebView2 dependencies and the four upstream license and notice files. The two module entries in its seal identify the pinned executables that the enrolled service can retrieve. The build checks the SharpSnmpLib and RustDesk publishers. Readiness inventories the PE files in both MSI tables and checks their signatures, including WebView2. The MSI must be smaller than 30,000,000 bytes. The manual production lane checks the signed bytes, timestamp, publisher and catalog before it writes release evidence.

Earlier agents use the 1.28.0 bridge from `bc82f05d`. The portal uses the retired Lite and Full manifest records to serve the signed 1.28.0 media until S4. Production signing rejects both records. The signing manifest's rollout gate is closed.

Pull-request upgrade tests rebuild 1.28.0 from that revision. To test the released modular Lite media, dispatch **Windows agent** with signing run `46853180799` and the prefilled artifact, MSI path and SHA-256. Both upgrade jobs verify the signed predecessor and its adjacent execution cabinet before installing it.

When regenerating the private candidate allowlist, update the version pins in `Test-PrivateAcceptanceCandidate.ps1` together. They currently require Agent 1.29.0, MSI 1.29.0.0 and Companion 0.1.22.

## Historical release instructions for 1.27.0 and Companion 0.1.21

The [SYSTEM delivery release record](../../docs/WESTY_NATIVE_DELIVERY_RELEASE.md)
allocates Agent 1.27.0 / MSI 1.27.0.0 / Companion 0.1.21 for the integrated native
changes since signed 1.26.24 / Companion 0.1.20. These include hello v2 and one-time
token rotation, the LAN deployer, SYSTEM shell work and Companion connection,
held-poll and action/screenshot changes. The Codex execution runtime stays at 0.160.1.

Use the unchanged normal `sign-release.yml` workflow after final PR and main CI.
Verify the signed media, source-inventory binding, versions and payload inventory
before publication; this workflow does not emit source archives. The portal and
realtime backend must both accept hello v2 before any 1.27.0 installation is offered.
The realtime deployment belongs to the coordinator and remains a separate prerequisite.
Keep `lan_deploy.enabled` off. The approved rollout uses the existing automatic-update
policy and preserves device holds; 8WV-FRANKIE (tenant 1 / agent 4) is the optional
first device. Signing, publication and installed acceptance remain separate evidence.
Historical private allowlists and receipts below are not the admission path.

## Historical 1.26.20 source preparation

The [Cua release handoff](../../docs/WESTY_CUA_INTEGRATION.md)
records allocated Agent 1.26.20 / MSI 1.26.20.0 / Companion 0.1.16, its historical
Lite/Full payload inventory and the remaining native/signing checklist. Use the
normal `sign-release.yml` path established by the
published 1.26.19 release.
Final source and package evidence await the remaining remote integration.
Historical private allowlists and receipts below are not the admission path.

## Historical signed private package: Full 1.26.18

Version 1.26.18 is the
browser-address and pointer-confirmation correction. It retains the
private 1.26.17 source scope and changes only those two repairs and the required
version bindings. No backend deployment, additional diagnostic round or new
backup is part of this patch. Signing run `38077424018` succeeded; MAIN verified
the downloaded signatures, source archives and all 11 packaged payloads. The
four temporary authorization fields are closed again. Frankie will download
the private GitHub artifact, install it on the
laptop and test it. MAIN has not delivered or installed it and stops after
closeout; installed acceptance remains pending.

## Previous private candidate: Full 1.26.17

Version 1.26.17 covers the
reviewed typing, launch and control-bar repairs, paired backend deployment,
fresh connection evidence and outstanding installed acceptance. The immutable
native candidate is `bae174d40683238b9841c6bcec974b5d45d3c2d0`. Private signing
run `38035081595` succeeded on 2026-10-10 at 07:41:46 UTC from trusted main
`bca25a5dd750c8c59a68c9c74de00de2f8a92699`. MAIN independently verified the
downloaded MSI, signatures, source archives and all 11 extracted payloads.
The accompanying policy closes the four temporary authorization fields; every
other source and trust pin is preserved. Installation on 8WV-FRANKIE succeeded
at 2026-10-10 07:54:25 UTC with no reboot and preserved identity/configuration.
Actual Westy browser and Notepad tests failed on 2026-10-10: navigation reached
Example Domain but did not follow its link, and Notepad remained blank. Both
tasks released control automatically. The next correction is private 1.26.18; no fleet
rollout is authorized.

## Historical corrective candidate: Full 1.26.16

Frankie's installed Full 1.26.15 failed desktop and browser acceptance: Chrome
did not launch, and Notepad opened but the requested work did not complete. The
new closed private packet binds Agent **1.26.16**, Companion **0.1.12** and Full
**1.26.16.0** to native source `5ee83951ef8c7df21cecba0027513483c46d4246`,
derived directly from installed `93cfa3dd2703e2795b5bab219fa935c957373e26`.

The two corrections preserve the authenticated parent capture-start time when
an isolated UI Automation reader returns an observation, and resolve a bare
executable name from the actual image of a matching window process in the fresh
inventory and the same Windows session. Explicit executable paths and ordinary
CreateProcess fallback remain supported. Observation expiry is unchanged;
capture completion does not renew an old view. Stop, Take control, action
history and one-shot execution remain in force.

The incremental change from installed `93cfa3dd` is exactly **12 native paths**:
the two fixes, their focused regressions and five version lines. The complete
review inventory remains anchored at `d749cd03` and contains **22 native paths**
and **five ancestry records**, preserving the previous read-isolation and
connection-recovery fixes. Unrelated employee-access and backlog features are
outside this installer source cut.

Milepost backend source remains `d749cd03674e7a13982296f28c5155f323fd67e4`.
The paired Safeharbor source remains `a357c91748384750d15c40650805db2c5d6e22e3`,
with its existing six-path review from `c0bab890`; this correction contains no
backend or Safeharbor changes. Existing provider, runtime and owner-approval
evidence retains its original source identity and actual timestamps. A receipt
for native `93cfa3dd` does not attest to the new `5ee83951` candidate.

The existing admission verifier retains independent source, ancestry, inventory
and canonical-archive pins; signature, timestamp, payload, identity, main-head,
backend-review and private-repository checks are unchanged. Linux runtime pins
use exact LF Git blobs; Windows signing archives use canonical CRLF and remain
separate evidence. Actual production-code regressions reproduce both failures
against the previous source and pass against this candidate using owned hidden
fixtures. They do not establish laptop acceptance.

The native source archive SHA-256 is
`c9146dac89d55e89e6f79161de2d5dc2e106c8a245843e99a9aec7561006c937`.
Closed policy checks passed 246 cases in each of PowerShell 7 and Windows
PowerShell 5.1; 122 affected repository checks passed. The exact source,
ancestry, inventory and archive checks passed independently.

The packet starts with `signingAuthorized=false`; `executionApproval`,
`backendReadyReceipt` and `expiresAtUtc` are null. The release owner must review
the new candidate against the genuine unchanged runtime evidence before opening
the existing main-committed execution window. Signing, delivery and working
laptop control remain pending. Milepost remains private. The accepted backup,
Frankie-owned installation/acceptance, held MP610/SH181 work and unknown job4446
remain unchanged. The later Notepad click with an unknown result after
`native_stop` remains unreplayed and its origin is not attributed. The sections
below retain historical receipts and their original sources and timestamps.

For the preceding Full 1.26.15, private signing run 38014012325 succeeded,
the package was independently verified and delivered, and PR674 closed the
execution window. Frankie then reported failed browser and Notepad acceptance.

## Files

| File | Purpose |
|---|---|
| `signing-manifest.json` | Explicit, wildcard-free classification of every artifact and how it is signed. |
| `signing-receipt.schema.json` | Credential-free receipt format; written only after full verification. Production receipts must carry non-null timestamp evidence; Test receipts may leave it null. |
| `MilepostSigningPolicy.psm1` | Import-safe, side-effect-free policy module — the SINGLE implementation of digest-evidence parsing, timestamp-evidence parsing, cert-store sign arguments (`/sm`), and manifest enforcement. Both the signing tool and its unit tests call it. |
| `MilepostSigningPolicy.Tests.ps1` | Deterministic unit tests for the module (no certificate, no signtool, no network). |
| `Invoke-MilepostAuthenticode.ps1` | The signing tool — `Plan` / `Test` / `Production` / `Verify`. |
| `Test-AuthenticodeReadiness.ps1` | Ephemeral, self-signed end-to-end proof. The only signing CI runs. |

## Verification is fail-closed on real evidence

- **Digest evidence (M1).** The signature digest is PARSED from `signtool verify /v` output (`Hash of file (<alg>)` / `Digest Algorithm: <alg>`) and normalized to uppercase. It is **never defaulted**: an absent digest, SHA-1, or any non-SHA256 value **fails** verification. The value recorded in the receipt is the value actually parsed.
- **Certificate store + `/sm` (M2).** The provider selects a certificate by exact thumbprint and **retains the store it was found in.** A `LocalMachine\My` certificate is signed with `/sm` (signtool searches `CurrentUser` by default); a `CurrentUser\My` certificate is signed without it.
- **Manifest enforcement (M3).** In `Production`, every artifact is matched — by its **canonical path**, never a caller-supplied role — against the committed manifest **before** any certificate lookup. Only an active first-party entry marked for a signing phase may be signed. Retired entries, third-party artifacts (RustDesk), `neverResign` entries, versioned copies, unknown/unclassified paths, ambiguous matches, and out-of-repo / traversal paths are all rejected.
- **Truthful receipts (M4).** `Production` requires `-ReceiptPath`; the receipt's timestamp is the **actual parsed TSA time** from verification (never `Get-Date`), and a required-but-unparseable timestamp **fails closed**.

Full design: [`docs/PHASE_1C_AUTHENTICODE_READINESS.md`](../../docs/PHASE_1C_AUTHENTICODE_READINESS.md).
Requirements and the historical client-by-client ruling (see the release-specific approval above):
[`docs/security/AUTHENTICODE_WIDER_ROLLOUT_GATE.md`](../../docs/security/AUTHENTICODE_WIDER_ROLLOUT_GATE.md).

## Modes (`Invoke-MilepostAuthenticode.ps1`)

- **Plan** — validate parameters and print what *would* be signed. No signing.
- **Test** — sign with an in-store certificate (e.g. ephemeral). SHA-256. Timestamp optional (the cert is
  disposable).
- **Production** — full fail-closed signing. **RFC 3161 timestamp mandatory.** Verifies every artifact.
  Never uploads or publishes. Refuses the byte-patched delivery path. (Not run in Phase 1C CI.)
- **Verify** — `signtool verify /pa /all /v` only.

## Providers

- **CertificateStore** — a cert in the Windows store, selected by **exact thumbprint** (includes a
  hardware-token cert). Requires Code Signing EKU + private key + in-date; unambiguous. **No PFX path, no
  password, no key export.**
- **ArtifactSigning** — Microsoft Artifact Signing (formerly *Trusted Signing*). Historical Phase 1C
  built the SignTool `/dlib /dmdf` argument plan only; the approved 2026-07-19 signing sprint added the
  fail-closed Production execution used by the manual workflow. Its metadata JSON holds only
  `Endpoint` / `CodeSigningAccountName` / `CertificateProfileName` / `CorrelationId` and **must contain
  no credentials**; authentication stays outside the repository.

## Phase 1D — policy manifest vs release evidence

This `signing-manifest.json` is **policy/classification only** — it lists filenames, party, and signing
policy, but has **no release-specific size or SHA-256**. Immutable enrollment delivery (Phase 1D) uses it
to authorize the core filename as a first-party installer. The runtime trust anchor is a
**separate release artifact evidence record** (`immutable-artifact-evidence.json`, generated by the
signing/release process) that carries the core filename, byte size, SHA-256 and signature evidence; the
delivery endpoints verify the actual installer against that record and stream it **byte-for-byte unchanged**.
`Test-AuthenticodeReadiness.ps1` emits + validates that evidence record's exact schema in CI. Production
delivers through the **immutable** mode with signed artifacts; `legacy` remains the code-default rollback.
Signing/evidence alone never grants rollout approval; see the release-specific authorization above.
See [`docs/PHASE_1D_IMMUTABLE_ENROLLMENT_DELIVERY.md`](../../docs/PHASE_1D_IMMUTABLE_ENROLLMENT_DELIVERY.md).

## Immutable-MSI rule (non-negotiable)

A signed MSI is immutable — **any byte changed after signing invalidates the signature.** The portal's
`download.php` byte-patches the `ENROLLKEY` placeholder into the served template, which is **incompatible**
with a signed MSI. Signed installers deliver enrollment via the existing MSI property instead:

```
msiexec /i EightWestAgent.msi ENROLLKEY=<64-hex-key> PORTAL=<url> /qn
```

Signing order: build agent → **sign exe** → WiX package → **sign MSI** → **verify** → versioned **copies of
the signed MSI**. RustDesk is third-party/vendor-signed and is **never** re-signed by 8 West IT.

## Local use (needs Windows + .NET SDK + WiX 5.0.2 + Windows SDK SignTool)

```powershell
# End-to-end readiness proof with a throwaway self-signed cert (cleans up after itself):
./agent/signing/Test-AuthenticodeReadiness.ps1

# Dogfood templates (unsigned — current default, unchanged):
./agent/build-templates.ps1                      # Core MSI, SigningMode None

# Validate the signing pipeline with your own in-store cert (Test signing; not for the portal path):
./agent/build-templates.ps1 -SigningMode Test -CertificateThumbprint <40-hex>

# Plan a production command without signing:
./agent/signing/Invoke-MilepostAuthenticode.ps1 -Mode Plan -Provider ArtifactSigning `
  -ArtifactSigningMetadataPath <sample.json> -TimestampUrl http://timestamp.acme/rfc3161 -Artifact <file>
```

`-SigningMode Production` requires the approved signing identity, timestamping and receipts.
Its output is exclusively for immutable delivery; placing it behind the legacy byte-patched
portal path invalidates the signature. A signing run does not authorize delivery or installation.

## Private companion acceptance lane

### Current 1.26.13 closed preparation

The [closed policy](private-acceptance-allowlist.json) now binds Agent **1.26.13**,
Companion **0.1.9** and MSI **1.26.13.0** to Milepost
`f068406c6e6f07df85d89f073384eee8e31776ea`, paired with Safeharbor
`d35c657a185e06d54d1012b87fe4fff8f0284a40`. These frozen cuts add the selected
branding and computer-clock changes, the control repairs in
[Milepost #656](https://github.com/Seckcey/8westit_webapp/pull/656) and
[Safeharbor #196](https://github.com/Seckcey/8_west_helpdesk/pull/196), and the
bounded Milepost fixes in [#654](https://github.com/Seckcey/8westit_webapp/pull/654)
and [#655](https://github.com/Seckcey/8westit_webapp/pull/655). Catalog,
employee-access, feedback/schema and unselected UID/cache/auth/JWKS/CI/private
work remain excluded.

The complete historical-baseline inventories contain **210 Milepost paths,
124 ancestry records and 29 merges**, plus **60 Safeharbor paths, 25 records
and seven merges**. Per-file hashes measure raw Git blobs; source archives use
the unchanged explicit `core.autocrlf=true` / `core.eol=crlf` contract. Linux
deployment artifacts and Safeharbor cache stamping require separate byte checks.
The receipt pins the reviewed new ICO while retaining the original avatar pin;
all source, payload, runtime, signature and compiled-icon checks remain in force.

Focused validation passed **233 policy checks in each of Windows PowerShell 5.1
and PowerShell 7**, plus **eight workflow checks**, including the unchanged
**47 payload** and **44 runtime** checks. The actual clean candidate passed the
current-main source verifier. These checks do not activate signing.

The candidate attestor is `codex:local:01a11f44-bfa1-7f62-bed3-8f41e3ccfffc`.
The planned Safeharbor schema observer is
`codex:local:01a11f40-8335-72d3-a8b5-a2b34b48b6e3`, a distinct role.
`signingAuthorized=false`; `executionApproval`, `backendReadyReceipt` and
`expiresAtUtc` remain null. Fresh runtime/readiness evidence, private signing
and delivery are pending. The agreed backend order is Safeharbor consumer first,
then Milepost producer, followed by private native signing and delivery; Frankie
owns installation. Rollback restores the previous Milepost projection before
reverting the Safeharbor consumer. Source verification does not establish
runtime, provider or physical acceptance.

### Latest delivered 1.26.12 private control-repair package

The delivered private lane bound Agent **1.26.12**, Companion **0.1.8** and MSI
**1.26.12.0** to frozen Milepost
`359a3a9df9e39bc2483a825d0da0056f8fd8db9c`, paired with Safeharbor
`e50ad5198d9267fb1fa469c7a303f365de2b6694`. The native candidate contains the
reviewed [PR #648](https://github.com/Seckcey/8westit_webapp/pull/648) repair on
frozen `03ef3a0f`, followed only by version literals, corresponding assertions
and status documentation. Safeharbor contains the seven
[PR #194](https://github.com/Seckcey/8_west_helpdesk/pull/194) paths on deployed
`74e36c17`. Then-current main's branding, catalog, clock, employee-access and feedback
changes are excluded from both candidates.

The complete historical-baseline inventories retain **177 Milepost paths,
118 ancestry records and 29 merges**, plus **48 Safeharbor paths, 22 records
and seven merges**. The exact single-deletion exception and absence checks for
both passive takeover files are unchanged. Independent checker constants bind
the new raw deltas, blob/mode/size inventories and canonical CRLF full/native
archives. Only literal candidate refs and the artifact name change in the
workflow; its actions, permissions, preflight, OIDC revalidation, concurrency,
payload/runtime/icon verification and private output rules are unchanged.

The app owners verified Milepost runtime `cc25a818` and deployed Safeharbor
`e50ad519`, restored the original report schedule and reviewed paired readiness
at **2026-10-09 05:03:46 UTC**. Material approval 62 retains its actual
**2026-10-08 16:19:48 UTC** decision; the attestor review is a separate event.
Existing provider results retain their original source and times; no AI-provider
request was repeated for this repair.

[Private run 37887789857](https://github.com/Seckcey/8westit_webapp/actions/runs/37887789857)
completed successfully at **05:19:49 UTC**, attempt 1, from trusted main
`6ff485e61a2fb02e37bbc6502714f1453e3d7606`. Artifact `11597217241` was
independently checked at **05:26:36 UTC**: the exact eighteen-file bundle,
three valid timestamped signatures, source archives and versions, all eleven
actual MSI payloads, upstream runtime/notices and compiled icons match.
The Full MSI is **114192384 bytes**, SHA-256
`2dfa3c65afc73ad0cdcb78991dd04057e53b94285c2452d7f3a2e20d7b508874`.

[PR #651](https://github.com/Seckcey/8westit_webapp/pull/651) restores the four
temporary fields: `signingAuthorized=false`; `executionApproval`,
`backendReadyReceipt` and `expiresAtUtc` are null. Every other policy value and
source/workflow/helper pin is preserved. The signed artifact retains the actual
authorization and readiness evidence. The existing laptop owner staged
`Westy-Full-1.26.12-37887789857.msi` in `C:\Users\FrankGonzalez\Downloads`
on 8WV-FRANKIE at **05:33:35 UTC**. Its independently rechecked size/hash,
timestamped signature and read-only MSI version match; the file was created
without overwrite and was not run. Frankie owns installation and live testing,
with the accepted backup retained. Physical control acceptance remains pending.

### Historical 1.26.11 browser and deliberate takeover delivery

[PR #637](https://github.com/Seckcey/8westit_webapp/pull/637) merged Agent
**1.26.11**, Companion **0.1.7** and MSI **1.26.11.0** from frozen Milepost
`03ef3a0facff47b1b40d0881306b46db6dc07db3`, paired with Safeharbor
`74e36c17942103227e6e6f144adfaaf6e9a921f8` (PRs #187 and #188). After the single
verified signing run, [PR #641](https://github.com/Seckcey/8westit_webapp/pull/641)
restores the four temporary fields: `signingAuthorized=false`; `executionApproval`,
`backendReadyReceipt` and `expiresAtUtc` are null. All other policy bytes are preserved.

The independently reproduced inventories bind 176 Milepost paths, 116 ancestry
records and 29 merges, plus 47 Safeharbor paths, 21 records and seven merges.
The only admitted deletion is the exact base-tracked `UserTakeoverMonitor.cs`;
both it and `TakeoverInput.cs` must be absent from Git and the checkout.
`TakeoverInput.cs` was added after the baseline, so its removal has no net deletion
record. The 28 backlog-board files are inventoried under their exact directory.
Independent source hashes, attestor identity, freshness, trust, payload,
manual-main and signing-concurrency checks remain in force.

Validation passed 216 policy assertions in Windows PowerShell 5.1, eight workflow
tests (including the unchanged 47 payload and 44 runtime checks), and actual clean
candidate/full/native archive verification. The 114 current-version guard tests
passed. The paired backend is deployed at Milepost `cc25a818ba03312d7dd0880b247db24904cf0d1f`
and Safeharbor `74e36c17942103227e6e6f144adfaaf6e9a921f8`. Actual provider,
service, actor, schema and cleanup evidence was reviewed at **2026-10-09 01:04:44 UTC**.
Material approval 62 and previous reviews retain their genuine times.

[Private run 37868845558](https://github.com/Seckcey/8westit_webapp/actions/runs/37868845558)
completed successfully at **01:20:02 UTC** from trusted main
`46eed352ab7ed1af9cc98c560fc00a4ab4ffafd8`. Artifact `11589533059` was independently
verified at **01:22:27 UTC**: all three signatures and timestamps, source versions
and archives, and all eleven actual embedded MSI payloads match their receipts.
The Full MSI is **114192384 bytes**, SHA-256
`e418aba17db8e3b021fbea0be18c9d78595cdd3092be7311759930ca46b53f89`.
The existing laptop owner staged `Westy-Full-1.26.11-37868845558.msi` in
`C:\Users\FrankGonzalez\Downloads` on 8WV-FRANKIE at **01:34:55 UTC**.
Actual staged size/hash, timestamped signature and read-only MSI version match.
The file was created without overwrite. Frankie owns installation and all
post-release tests; the accepted backup remains sufficient.
Cleanup owner acceptance passed on the prior package; browser/Notepad outcomes
and old unknown records remain unresolved without replay. No fleet publication
or physical acceptance is implied by private signing or staging.

### Historical 1.26.10 connection-repair admission

Owner testing of the signed 1.26.9 package failed connection accuracy and computer
tool availability and reported a later automatic disconnect. The source repair in
[Milepost PR #631](https://github.com/Seckcey/8westit_webapp/pull/631) and its
[cold-load correction #633](https://github.com/Seckcey/8westit_webapp/pull/633), paired with
[Safeharbor PR #185](https://github.com/Seckcey/8_west_helpdesk/pull/185), targets
Agent 1.26.10, MSI 1.26.10.0 and Companion 0.1.6. These versions do not inherit
the older candidate's admission, readiness observation or signing window.

The closed adaptation in [PR #632](https://github.com/Seckcey/8westit_webapp/pull/632)
pins Milepost `71b20143bed6760e0faeb70482e1f5a31890c519` and Safeharbor
`9c5e6b25728a2d4bb28ca8dcd52453155b1a506a`. Its complete inventories contain
145 Milepost paths, 96 ancestry records and 24 merges, plus 47 Safeharbor paths,
14 ancestry records and three merges. Independent checker constants and literal
workflow checkouts bind this exact pair. PR #632 kept all four activation fields
false/null. The worker passed 200 policy checks in each PowerShell runtime,
47 payload checks, 44 runtime checks, eight workflow checks and actual frozen-source
archive verification. Those checks do not supply current backend readiness.

Milepost deployment [37841233438](https://github.com/Seckcey/8westit_webapp/actions/runs/37841233438)
installed `44d441439433a3253f5938755f897697dfd32916` at 2026-10-08 20:41:22 UTC;
its tree matches the frozen Milepost candidate. The receiver changed one runtime
file, retained the prior file and release state for rollback, and completed its
normal graceful reload. Configuration remained unchanged and login returned HTTP 200.
Safeharbor's paired release `eb7d18515f2d801834b93dab85a06f602a3f4df4` is installed,
its original report scheduler is active, and configuration stayed unchanged.
The fresh root schema observation at 20:52:37 UTC verified the table and both
trigger definitions. Each backend passed exactly one provider request: Milepost
at 20:58:20 UTC and Safeharbor at 21:02:19 UTC. The separate authenticated browser
check at 20:56:56 UTC returned uncached HTTP 200 with tools enabled. Actor,
schema and cleanup checks passed; original migration receipt hashes matched.

[PR #634](https://github.com/Seckcey/8westit_webapp/pull/634) temporarily activates
only the four authorization fields after the assigned app coordinator's genuine
2026-10-08 21:10:33 UTC review, expiring at 2026-10-09 01:10:33 UTC. The new paired
evidence SHA-256 is `bdb044163437a45bebeee93113682f78459b5e76996e92ad45f4cf583d52bfe5`.
The source, trust, inventory, version, checker and workflow bindings are unchanged.
Genuine material approval 62 retains its original 16:19:48 UTC decision time.
Private signing [run 37846530197](https://github.com/Seckcey/8westit_webapp/actions/runs/37846530197)
succeeded from trusted main `396283319093a69657d27bbc10a278b173d4f935`.
The app coordinator independently verified downloaded artifact `11580202597`,
all three timestamped signatures, both source archives, the upstream runtime and
notices, RustDesk's vendor/pin, all eleven embedded payloads and the MSI/EXE icon.
The Full MSI is **114188288 bytes**, SHA-256
`0ec34c0d2b69d12a8d00518d27482b3c09efa7eb25f7aeddefe3db2361b4aafa`.
Its actual signer is `FF5D4BEA59F25BD48FF1CE2720C5B9C004B86614`.
[PR #636](https://github.com/Seckcey/8westit_webapp/pull/636) closes only the four
authorization fields to false/null after that verification. It preserves the
genuine earlier review and signing receipts. Laptop staging remains pending at
this checkpoint; no installer was executed. Backend readiness does not establish
laptop commands, control, Stop,
disconnect or alert acceptance. The prior unknown history and job 4446 are preserved;
Milepost is not claimed to be wholly idle.

The same implementation worker owns the exact new-source policy/checker/test
adaptation. The suite explicitly
assigned the current Milepost app coordinator to review and attest this new
candidate using fresh backend, provider, actor, schema and cleanup evidence and
its own actual review time. The app coordinators retain their respective backend
release duties; the existing laptop owner stages the independently verified
unchanged package. Frankie owns installation and all live post-release tests.
The accepted recovery backup remains sufficient. Genuine material approval 62
retains its original decision time if the approved material is unchanged.

The historical receipts below remain immutable. Preparing the repair, merging
source or passing synthetic checks does not activate signing or establish a
successful laptop repair. See [the connection-repair status](../../docs/WESTY_LOCAL_CONTROL.md)
for the source findings and remaining delivery evidence.

### Historical 1.26.9 candidate and signing

`sign-private-acceptance.yml` is a separate manual, main-only supply lane for
**8WV-FRANKIE**, not a release or installation workflow. The main-controlled
`private-acceptance-allowlist.json` defaults to `signingAuthorized: false`.
The 1.26.9 adaptation in [PR #628](https://github.com/Seckcey/8westit_webapp/pull/628)
pins documented Milepost `954d8f701f2e37be51b276c93635b4c5f3bf357d` and
Safeharbor `e9e3990c317d0229dcf624e7a538603a2f9810d4`, retaining the same
baselines below. It covers 144 Milepost files, 75 ancestry records and 19 merges;
Safeharbor covers 44 files, ten ancestry records and two merges. Independent
checker constants bind raw blobs/modes/sizes, deltas, ancestry, inventories and
canonical full/native archives. The native archive SHA-256 is
`979d2b422924be5cb6346b3401180a46b0b8f29e350d5a19e4739af3348f5636`.
The versions are Agent 1.26.9, MSI 1.26.9.0 and Companion 0.1.5.
PR #628 installed this adaptation with all four activation fields false/null.
[PR #629](https://github.com/Seckcey/8westit_webapp/pull/629) temporarily activates
only those fields after actual backend readiness. Genuine material approval 62
was recorded at 2026-10-08 16:19:48 UTC. Milepost and Safeharbor provider tests
passed at 16:37:57 UTC and 16:38:09 UTC; authenticated service, binding, schema
and cleanup evidence were verified separately. The root execution review is
16:41:24.5726385 UTC, expiring at 20:41:24.5726385 UTC, with evidence SHA-256
`80621bab653a2250f7a84ac813ae2c4cb2e63da175f15bc93e61bba5c3deb36c`.
The worker's 193 policy checks in each PowerShell runtime and eight workflow
checks passed. Source, trust, inventory and workflow bytes are unchanged.
Private signing run 37812644920 passed. The coordinator independently verified
the downloaded MSI, all three signatures and eleven embedded files; the actual
current signer is `FF5D4BEA59F25BD48FF1CE2720C5B9C004B86614`.
The verified file is staged in 8WV-FRANKIE's Downloads as
`Westy-Full-1.26.9-37812644920.msi`; it was not executed. PR #630 returns only
the four activation fields to false/null after the verified run. Earlier approval
and signed receipts retain their original timestamps and scope. Frankie owns
installation and live acceptance.

The earlier PR #626 candidate is superseded after the PowerShell startup
correction in PR #627. Full implementation run 37739704678 passed; the final
documented candidate retains the exact tested application bytes. The policy
rejects the previous candidate and backend attestation. The schema-proof helper
used the actual postdeployment root observation at 2026-10-08 16:23:17 UTC within
its original 30-minute validity window; that historical observation is not renewed.

Historical 1.26.8 schema-2 admission pinned Milepost `96a758c888bd324d0be1769437255d89f4808b2b`
against baseline `054210ee23b012eebfc807793c1643bba8faf363`, paired with Safeharbor
`1da4f750eb5aeb4581bddc96957fdca445132596` against
`e8009b62e9807296670f38727d4778f9d442bb51`. Trusted checker constants pin all 134
and 41 path/blob/mode/size/digest records, the complete reviewed multi-commit and
merge ancestry, raw deltas and full archives. The actual Milepost native archive
is separately measured. Exact review archive bytes use explicit
`core.autocrlf=true` and `core.eol=crlf`; Git blob hashes retain original bytes.
The admitted versions are agent 1.26.8, MSI 1.26.8.0 and companion 0.1.4.
All 52 Milepost ancestry records, including thirteen merges and intervening signing
policy repairs, are retained; Safeharbor includes six records and one merge.
The earlier 1.26.7 candidate `8b3799ff`, 1.26.6 candidate `ae18462e` and
`a0b53d50` over `e68b28ab` fourteen-file candidate are historical;
their receipts are not rewritten or reused as this candidate's acceptance.
Public targets, pins and delivery remain unchanged by this lane.

Historical 1.26.7 private run [37681533788](https://github.com/Seckcey/8westit_webapp/actions/runs/37681533788)
succeeded, and the coordinator independently verified the downloaded artifact,
source archives, signatures and all eleven MSI payloads. The historical 1.26.8 source
adaptation was initially merged with all four activation fields at false/null.
The coordinator reviewed a private execution window from
2026-10-08 02:04:49.1071552 UTC through 06:04:49.1071552 UTC, supported by retained
paired-backend evidence SHA-256
`8eeda0701ec5499591165ff485a4bb389fdc4908cafac4bf0e070d256629a900`.
Both backend updates are deployed, and their actual provider, binding and cleanup
checks passed. The unchanged original staff material approval remains current;
this execution review is not a new human decision. Only the four activation
fields change. Private run [37718271692](https://github.com/Seckcey/8westit_webapp/actions/runs/37718271692)
now succeeded from trusted main `921c01dd396585cc168bfef299b013a113177094`, after
its normal CI passed. The coordinator independently verified downloaded
artifact `11524876978`, all three timestamped native/MSI signatures, source
archives, runtime/notices and all eleven embedded MSI payloads. The Full MSI is
114159616 bytes, SHA-256
`d8df4fab038abac124b54c6a7071b9111af66be98aa861420b637782a68f7400`.
The four activation fields are returned to false/null after this run; genuine
review timestamps remain in the artifact receipt and history. Source and trust
guards are unchanged. Frankie accepted the existing backup and owns laptop
installation and testing; those outcomes remain unverified by the coordinator.
The original 1.26.7
2026-10-07 20:06:01 UTC execution
review, 2026-10-08 00:06:01 UTC expiry and 19:58:42 UTC backend verification remain
in the signed-run receipt and Git history. Those records do not authorize 1.26.8;
the current source pair uses the separately retained evidence and review above.
See the complete contract above for the verified artifact identities and separate
CI, staging and user-owned installation status.

As inspected on October 4, GitHub reports no required-reviewer/environment branch
policy on `milepost-signing`, no main branch protection, and no repository rulesets.
The coordinator explicitly retains reviewed, main-committed authorization plus
manual dispatch as the available control. This is **not an enforced GitHub reviewer
gate**. Do not bypass a configured rule if one is later added. This lane changes no
environment policy, Azure federation, account, certificate profile or trust store.

Before any execution, the coordinator must separately review the workflow and
exact candidate, confirm backend readiness and the owner-approved recovery scope, and
approve a main-committed execution receipt. Activation requires an explicit boolean,
reviewer/reference/time, a closed backend attestation from the assigned coordinator and an expiry at most
24 hours after approval. Backend attestation pins the exact pair, assigned reviewer's task identity,
actual UTC verification less than 24 hours old, and an opaque matching SHA-256
evidence reference. It is a server-readiness attestation, not a fabricated human
approval or independently fetched live proof. Actual backend source/schema,
provider/cleanup/service health and current staff AI-material approval precede
signing; installed signed endpoint execution acceptance follows it. On October 7,
Frankie accepted the successful 1.26.5 backup capture, waived separate backup
verification, and took ownership of installation and the later live checks.
Those remain user-owned outcomes and are not additional assistant signing gates. No circular
installed-v2 prerequisite or separate command-response signer is introduced.
Dispatch requires the exact current main SHA, exact candidate SHA, and
`SIGN PRIVATE 8WV-FRANKIE ONLY`. Preparing or merging the disabled lane grants none
of that authority. Never enable it merely to exercise CI.

The preflight job has only read access. The signing job revalidates the receipt,
live main head and candidate before requesting the unchanged environment's OIDC
identity, again before building, and before retaining output. The shared
`milepost-release-signing` mutex serializes both lanes. The builder uses Production/ArtifactSigning and the exact reviewed candidate. Both native peers require valid timestamped signatures from the same certificate.
Trusted main reads the closed table and stream inventories, verifies the single cabinet, compares all twelve packaged files to their build inputs, and checks the four notices and the reviewed icon inputs.

One seven-day Actions artifact contains the verified core MSI, native executables,
signature receipts, full/native source archives and private provenance receipt. Repository-private
access is not a cryptographic device lock. It supplies no release, tag, target, pin,
server transfer, installation, trust change or reboot. The agreed release and
laptop owners retain the separate unchanged-byte staging handoff; Frankie owns
installation and live testing. Preserve the independently verified signed
Full rollback MSI for the actual installed predecessor and protected laptop-local
identity/configuration. Failed MSI transaction
rollback does not authorize post-commit removal/reinstall or automatic downgrade.

`PrivateAcceptancePolicy.Tests.ps1` and the Node workflow tests exercise denial of
wrong/expired authorization, main drift, changed parents/blobs/modes/path inventory,
mutually changed policy/delta, stale or foreign backend attestations, untrusted
signatures, missing timestamps, mismatched native signers and altered runtime/notices/icons. They create
no certificate and perform no build, login, signing or installation.

The committed authorization can be disabled with null execution fields or enabled
with a reviewed receipt and a positive window of at most 24 hours. CI validates
that structure and calls the real policy helper at a synthetic time inside the
recorded window so historical checks do not expire. Separate refusal fixtures cover
disabled, incomplete, future, expired and overlong authorizations. Actual dispatch
continues to use genuine UTC time; passing CI does not authorize signing or extend
the recorded window. The coordinator closes the authorization after the reviewed run.
Authorization timestamps use explicit ISO UTC instants. The checker preserves UTC
when PowerShell deserializes them as typed dates, rejects ambiguous local dates,
and parses strings with invariant culture. Both PowerShell 5.1 and 7 fixtures cover
the exact approval/expiry boundaries without changing the host timezone or culture.

## Never

- Never commit a certificate, private key, `.pfx`/`.p12`/`.snk`/`.key`, signed MSI/EXE, receipt, or signing
  log. `.gitignore` covers the key material and build output.
- Never re-sign a third-party binary (RustDesk keeps its vendor signature).
- Never upload or publish a signing output from ordinary test-only CI. Authorized manual signing
  workflows may retain their explicitly verified private Actions artifacts.
- Never claim signing opens a delivery or installation gate.
