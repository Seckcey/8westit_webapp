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
build scripts, the two native CI compiler versions and release config helpers. It leaves `go 1.21`, Go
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

The current portal source `caa432e3fc2f798fd028b9af90800ea670c0bded` contains
exactly the same complete agent directories as the bound published releases.
Its agent and release-tool inputs also match base `5745bbb`. The existing builders
can therefore produce a separately qualified release set from `caa432e3` with an
explicit Go 1.26.10 environment, naturally satisfying the deployed-SHA condition
without a portal deployment. This release set and the future compiler-pin PR have
different provenance and must retain their respective source identities.

Later release-tool commit `4f52ceb4175cdc75430046c5f62b4af63535746e` is retained.
Its `tools/native-release/config_pins.php` helper changes only literal pin values,
preserves includes and unrelated config bytes, then proves the loaded result.
Linux's current renderer sets `enabled=true`; the named executor must establish
the existing live value remains true rather than authorizing a flag change. Mac's
renderer requires the existing enabled value to be literal true and only changes
the two hashes when no Companion bundle is supplied. No Companion is rebuilt here.

**Both public channels must stay consistent.** The current configuration also has
`native_agent_management.releases.{macos,linux}.{amd64,arm64}` tuples for these same
files. At the base revision, the ordinary Linux and Mac renderers explicitly prove
every other loaded configuration value is unchanged, so they cannot update these
parallel tuples.
`portal/public/api/native_update.php:16-31` opens and verifies the artifact against
the native tuple before signing a manifest or returning artifact bytes.
`portal/lib/native_update.php:39-41` requires exact size and SHA-256. Replacing
ordinary installer bytes while retaining the old native tuples would therefore
return HTTP 503 for both native manifest and artifact requests. Ordinary-only
publication is not a coherent release.

This repair extends each existing platform renderer and its `check-config`
expectation to update both ordinary pins and the already published native
platform's `sha256`, integer `size_bytes` and `source_commit` leaves. Native
versions and Linux package versions must already match the rebuilt release;
versions, artifact paths, enabled flags, pilot membership, keys, unknown fields and
the opposite platform are preserved. An absent native channel or platform stays
absent. The text helper resolves one unique top-level native block followed by
direct-child keys, supports literal `[...]` and `array(...)`, and replaces only
existing whole string/integer literals. It does not impose a root-return layout,
evaluate the config for token inspection, or freeze includes.

Read-only token inspection as the actual Milepost service principal confirmed all
four live tuple paths are unique literal arrays in the current config file, with
string-literal hashes/source commits and integer-literal sizes. No raw config,
tokens, values or key metadata were exported by that inspection.

The existing publication sequence remains Linux prepare/validate/publish, followed
by Mac prepare/validate/publish against the now-current Linux config. Each existing
publisher renames both platform artifacts before its one final config rename;
that config commit now changes ordinary and native pins together. Preparing both
stages against the old config would correctly make the second stage stale. The
final four-target state must be independently read back. No publisher, lock,
runtime API, CLI, channel, automatic update or signing policy is changed.

The existing `tools/native-release/prepare-config.php` does not support the current
release as a normal input: it hardcodes Mac 0.5.0 at lines 21 and 101, hardcodes
pilot membership at lines 90-91, reads the existing private key at line 83, signs
manifests at lines 64/111, and requires the new artifact bytes already published at
line 110. Its whole-config `var_export` at line 119 would freeze included values.
The current literal pin helper only handles string/boolean leaves in one named
block; it supplies no supported nested release-tuple/size update operation.
The legacy preparation tool is not invoked by this repair. The existing ordinary
renderers can stage metadata coherently without a publication-time private-key
read or manual signature operation. Focused synthetic tests use temporary fixture
keys to verify the unchanged manifest/open/sign contract. They do not invoke an
endpoint or use production signing authority. The expanded PR is limited to eleven
explicitly owned files, including its focused tests and this note.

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

Offline inspection of the actual inventory copies adds a narrower signature fact:
current public amd64 has no `LC_CODE_SIGNATURE`; arm64 has one CodeDirectory with
flags `0x20002` (ad-hoc/linker-signed), identifier `a.out`, 1,638 valid SHA-256 page
hashes and no CMS signature slot. This matches Go's ad-hoc linker format, not a
Developer ID CMS signature. No macOS trust or notarization-service test was run.
New release candidates must be compared with this actual structure; historical
documentation using different artifact hashes is not current signature proof.

## Retained module defaults and the included fix

The Go 1.26.10 source applies the distrusted-SPKI filter to all otherwise valid
pure-Go candidate chains in `crypto/x509/verify.go`, and separately to chains
returned by the macOS verifier in `crypto/x509/root_darwin.go`. Neither check nor
the shared helper has a GODEBUG/module-version opt-out. The official
`internal/godebugs/table.go` has no denylist opt-out setting. The retained `go 1.21`
defaults therefore do not disable GO-2026-6809. Qualification also retains actual
compiler-source hashes and executable metadata to bind this conclusion to the
built release set.

Legacy HTTP/cookie/parser defaults remain outside this repair's mitigation claim.
The native production Go sources do not expose `net/http` servers, ServeContent or
ReadRequest handlers; their local IPC uses Unix sockets, and portal clients have
no cookie jar. This is not a claim that every client parser behavior is unaffected,
and does not import a separate HTTP-server policy or justify a module-language bump.

After separately authorized publication, technical readback must compare the
ordinary public installer bytes, configured pins/source tuple and all embedded
compiler records with the admitted final artifacts. Published files, server
manifest signing and installed-endpoint acceptance are separate evidence.

## Status

Source repair prepared. At pre-coherence commit
`5fb655a7d77ff389e22b16ec9a19891840945feb`, all seven PR checks passed, including
native Linux and macOS CI. The expanded coherence candidate requires fresh
exact-head CI and focused synthetic publication/signature-contract proof. Coastline artifact
qualification, integration and coherent public publication remain pending. No
published or installed artifact has been changed by this source repair.
