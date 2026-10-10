# Private Westy Full 1.26.18

Status: signed private package ready for Frankie to download and test. MAIN
has not delivered or installed it on the laptop; live acceptance is pending.
The target remains only 8WV-FRANKIE.

This patch contains the current browser-address and pointer-confirmation fixes:

- A complete ordinary browser document takes priority over unfocused browser
  address fields. Actual controller documents and incomplete observations retain
  their existing handling.
- Pointer markers fit within the 32 bits preserved by the observed Windows
  mouse path, allowing delivered clicks to retain their confirmation. Partial
  or unknown delivery remains truthful; uncertain clicks are not replayed.
- Failed pointer batches close before diagnostic logging. Existing approved
  failure records retain bounded, content-free cause information.

Frozen worker sources are browser `3e30401592709ba4a32beea61d521b8c6809a8c4`
and pointer `76aa940d907b72b74276e38a915aaf0454ed95f1`. MAIN mechanically combined
them as `411deb20894e84d93781eb7293f02fc318ad1ea9`; both diagnostic methods were
preserved by the automatic merge. Selected private source is
`6ff48db4f5baf8e2a2baadb01e78bc820c490f52`, based on installed private17
`bae174d4`. It contains 18 incremental paths; the cumulative review from
`d749cd03` contains 37 paths and 11 parent records. Agent is 1.26.18, MSI is
1.26.18.0 and Companion is 0.1.14. Normal controls `00ea68ec` were mechanically
integrated as `aacb4a3b`, with exact runtime, installer and affected native-test
equality to the selected source.

Existing hosted launch check `38075902951` exposed a missing BrowserAddress
compile link in the peer fixture. The one-line correction and updated source
pins (`8b8c7c97`, `d7037c5f`) were integrated as `419ded95`, `576a3b4f`.
The fixture then built with no warnings or errors. Product runtime blobs are
unchanged by this correction; no new test case or tooling was added. The normal
branch retains its earlier standard-user `Test-ServicePeer.ps1` harness.

MAIN independently reproduced the full source archive
`8f871d1a2a9e30a59e6a692aae428def695127891274985b6fe3510f8ef21d66`
and native archive
`68f3326e9f56915ed38e6610c83e3a257eaa82cff3c519e40bcfdf280f060435`.
Existing package builds succeeded; existing release fixtures passed 246 policy
and 122 repository checks. No new test cases were added during packaging.

The actual MAIN candidate review at 2026-10-10 18:34:57 UTC binds this source to
the unchanged deployed Milepost `4f0cab0f` and Safeharbor `4b1ff4fd`. Private
attestation SHA-256 is
`b4bc27edc5e768286aadc38d03a854c651335a7558c2c4019606a9293874aee4`.
It retains the genuine provider observations at 07:18:49 and 07:21:05 UTC and
schema observation at 07:18:14 UTC. These were not rerun or retimed; the schema
proof's short freshness condition was satisfied in the original invocation.
Material approval 62 remains dated 2026-10-08 16:19:48 UTC. The operator signing
window is 18:34:57-20:27:26 UTC under existing owner authority, not a new human
approval. The four existing activation fields were temporarily opened for the
successful signing run and are closed again in the accompanying policy.

Existing evidence includes 373 browser contract assertions, 41 pointer
confirmation assertions, 64 pointer boundary assertions and clean native
builds. The original source reproduces both corrected source defects. The
local Windows marker observation is separate from laptop acceptance.

The single read-only laptop browser probe already completed before the owner's
hold arrived. Its 11:14:37-38 PDT snapshot classified the Example Domain window
as available and the controller window as excluded under both versions. It did
not reproduce the earlier browser failure or establish that the browser fix
resolves it. No additional probe or live task was run after the hold.

The owner directed no additional checks, tooling or manual test rounds. MAIN
will finish this patch through the existing private release process, then stop
until Frankie responds. Frankie will download the signed package from private
GitHub on the laptop, install it and run the live tests. MAIN will not deliver,
stage, install or launch it on the laptop. The accepted backup remains sufficient, unknown job
4446 and earlier uncertain clicks remain untouched, and other development stays
on hold. No fleet publication or broader release is authorized.

## Signed artifact and owner download

PR [686](https://github.com/Seckcey/8westit_webapp/pull/686) merged normally as
`1765f4f52ac5da9f92a056ff74876ff08f3a29e8` on 2026-10-10 at 11:50:29 PDT.
The merged tree exactly matches the reviewed PR head. Existing Milepost CI
`38076388693`, Windows launch `38076388617` and mobile `38076388677` passed.

Private signing [run 38077424018](https://github.com/Seckcey/8westit_webapp/actions/runs/38077424018)
succeeded for that trusted main and selected source `6ff48db4`. The private
artifact is `11678903125`, 278,835,619 bytes, with GitHub SHA-256
`88bff88d0d0a90d527f0461c0831c59ea5d64bdfaff23e32e9b1ba6d376091f9`.

[Download the private 1.26.18 ZIP](https://github.com/Seckcey/8westit_webapp/actions/runs/38077424018/artifacts/11678903125)
while signed into the authorized GitHub account. Extract the ZIP and run
`agent-template-full.msi` on 8WV-FRANKIE. The installer reports Full 1.26.18.0;
the package contains Agent 1.26.18 and Companion 0.1.14. Artifact retention ends
2026-10-17 at 11:54:18 PDT. The repository remains private.

MAIN independently verified the downloaded x64 MSI, native product/source
versions, all three valid timestamped 8 West Ventures signatures, both source
archives, the pinned runtime and all 11 extracted payloads. No payload was run
or installed during verification. Signer thumbprint is
`C8C4C3CFDC63199A463BB9F0EC8F534B09AEF4CE`.

| Artifact | Bytes | SHA-256 |
| --- | ---: | --- |
| agent-template-full.msi | 116,932,608 | `d0cd9bab405d478640cd2f113c24f6768384dd71291e6a72c55f78ad467075ea` |
| EightWestAgent.exe | 530,744 | `90aa6842cfa17d2c59bb6d601f008e6174bef0d4e73df11289a60476d4fc972a` |
| WestyDesktop.exe | 2,010,936 | `385175c1dae5a949156b622bd0a001aeb4b918925b18ca057c9751a6565827b3` |

The closed policy SHA-256 is
`e9489a3ba169edcc5cc606a0e07fb1aec1cb2a2dd83f5c29a8c437b8079e66bb`.
Closure changes only signingAuthorized, executionApproval, backendReadyReceipt
and expiresAtUtc; all source and trust pins remain unchanged. No backend release
or fleet publication accompanies this native patch.

Frankie owns download, installation and live browser/Notepad acceptance. No
laptop staging, process stop, installation job, launch or acceptance was run for
1.26.18. The unbound delivery template remains unused. Work stops after release
closeout until Frankie responds; successful signing is not a claim that the
reported laptop failures are resolved.
