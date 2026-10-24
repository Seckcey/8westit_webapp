# Native Go security rebuild — October 23, 2026

## Reason and source boundary

[GO-2026-6809 / CVE-2026-111943](https://pkg.go.dev/vuln/GO-2026-6809)
affects `crypto/x509.Certificate.Verify` before Go 1.26.10 (and Go 1.27 before
1.27.3). It adds protection against specific distrusted intermediate certificates
in cases where the platform trust store has not already been updated. This is
compiler applicability evidence, not evidence of exploitation or an affected
endpoint trust store.

The October 23 inventory inspected byte-exact copies of the existing public
installer files using `go version -m`, without executing an agent. All six
executables embed Go 1.26.5:

| Published release | Bound source | Published SHA-256, amd64 / arm64 |
| --- | --- | --- |
| Linux agent 0.2.4, Debian package 0.2.4-1 (agent and helper) | `7596156905c6794b11590b55bb6bae57647997ab` | `ed61486ca6d778c5d5bbfdb88285f34f2f5c16e9b208a390b850cfa08e8a7a42` / `9350c4e4078071c0d2fc871ef88c3295395532344e1165f8101f78f9b34a7183` |
| Mac agent 0.6.0 | `837488081778d7b778861f39103f11f4a0511e9b` | `ba133a0f452d235993071ee0d0f1261f5e138397d1f45ddcf2e428ca175add74` / `c3fde0d347612710dedd5c27dd3aa9a40b4fdf67f790c1571f3a04fa8d389ab5` |

Linux source binding comes from the configured source commit and package hashes;
its executables omit VCS metadata. Mac executable VCS revisions match the stated
source, with `vcs.modified=false`. Both ordinary delivery flags were already true.
Both released portal clients use normal HTTPS verification; this repair preserves
their transports and application behavior.

At base `5745bbb766b098a74232925a9abdeb4234802e94`, both complete agent source
directories match their respective published source commits. The repair changes
build scripts and the two native CI compiler versions. It leaves `go 1.21`, Go
application source, dependencies, package/version contracts, feature defaults,
delivery flags, signing authority and endpoint activation unchanged.

## Compiler and engineering qualification

The three build entry points require the actual local compiler `go1.26.10` and
export `GOTOOLCHAIN=local` to prevent ambient automatic toolchain selection. Each
built agent/helper is checked with `go version -m` before admission to the release
bundle. Mac's existing OS/architecture/module/VCS checks remain in place. Native
CI uses 1.26.10 with its existing test commands and action pins.

Release tuples remain Linux `0.2.4` / `0.2.4-1` and Mac `0.6.0`. New source-bound
release manifests and SHA-256 pins identify the compiler rebuild. Reusing these
versions does not establish that an installed endpoint was updated, and is not an
instruction to reinstall or activate an update.

Qualification must record the exact candidate commit and Go toolchain provenance,
run existing unit/race/vet checks, build both OS/architecture pairs plus both Linux
helpers, inspect packages and all six compiler records, and bind the bundle hashes
to that candidate. Cross-building Mac on Linux does not execute Darwin-only tests;
the existing native macOS CI supplies that separate evidence. The focused regression
test exercises stale compiler rejection before output creation and mismatched
embedded compiler rejection. Its synthetic fixtures are not release artifacts.

Container qualification runs only on Coastline, in a unique task directory/container,
after the release lead grants the queue slot and the worker holds the existing
canonical `/home/seckcey/.local/8west-validation/heavy.lock` nonblocking descriptor.
The worker removes only its own containers and releases its descriptor afterward.
No desktop Docker, endpoint agent execution, private fleet, signing or key access
is part of this qualification.

## Existing publication path and remaining gates

The existing `tools/{linux,mac}-release/prepare-stage.sh` paths validate the bundle,
render a private staged config and retain base/staged config hashes. Their
`publish-stage.sh` paths require the protected deployed SHA to equal the bundle
source, acquire the shared operation lock and revalidate both optimistic locks.
Both artifacts are renamed before the config pins are atomically renamed last.
Production bundle validators deliberately do not require a Go installation.

Later release-tool commit `4f52ceb4175cdc75430046c5f62b4af63535746e` is retained.
Its `tools/native-release/config_pins.php` helper changes only literal pin values,
preserves includes and unrelated config bytes, then proves the loaded result.
Linux's current renderer sets `enabled=true`; the named executor must establish
the existing live value remains true rather than authorizing a flag change. Mac's
renderer requires the existing enabled value to be literal true and only changes
the two hashes when no Companion bundle is supplied. No Companion is rebuilt here.

The existing publication scripts unconditionally create immediate rollback copies
of the live config and artifacts: Linux `publish-stage.sh:91-100`, Mac
`publish-stage.sh:96-110`. The batch accepts existing backup material and excludes
new pre-update capture. That conflict is a release-lead decision before running
these paths; this repair does not bypass or rewrite them. Their existing rollback
directories and publish receipts describe the prior artifact/config tuple. Any
rollback must respect concurrent unrelated config changes and the shared lock.

Publication also requires normal PR/documentation review, exact-head CI, the
agreed integration and deployment owner/sequence, reconciliation of all intervening
portal changes required by the deployed-SHA gate, and verified rollback material.
The accepted post-publication capture must use the established scoped route.

Go build metadata does not prove Apple signing or notarization status. Cross-built
Mac output is an engineering candidate only; it must not overwrite a signed or
notarized public artifact without the same required signature policy being met.
An existing signing owner must establish that policy and reserve any required
signing operation. The existing server Ed25519 manifest mechanism in
`portal/lib/native_update.php` remains unchanged. This worker does not read keys,
sign, generate keys, publish, change rollout flags, or invoke endpoint updates.

After separately authorized publication, technical readback must compare the
ordinary public installer bytes, configured pins/source tuple and all embedded
compiler records with the admitted final artifacts. Published files, server
manifest signing and installed-endpoint acceptance are separate evidence.

## Status

Source repair prepared; candidate build, full native CI, integration and public
artifact publication remain pending. No published or installed artifact has been
changed by this source repair.
