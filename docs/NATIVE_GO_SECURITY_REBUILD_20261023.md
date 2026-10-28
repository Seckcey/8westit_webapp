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
pre-rebuild executables embedded Go 1.26.5:

| Pre-rebuild release | Bound source | Pre-rebuild SHA-256, amd64 / arm64 |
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

The shipping set, published on October 24, was built and qualified from the
unchanged deployed source `caa432e3fc2f798fd028b9af90800ea670c0bded`:

| Published rebuilt artifact | Bytes | SHA-256 |
| --- | ---: | --- |
| Linux amd64 Debian package | 2,605,532 | `b0305949c218b67eb4a1cb923baf3faaf1fb94ba761eddd64ad3482b82062fbe` |
| Linux arm64 Debian package | 2,252,360 | `ceb915be2f31f151cacb075b931b55314ea64f7e6280dd83e0e9f721e28d677e` |
| Mac amd64 | 7,328,496 | `a66de69dfeb41dcb133776629c5303a9a9d82d75098b9ed9d1b7ee5b89240bce` |
| Mac arm64 | 6,795,106 | `57665418cc857d45b942e814c974546ba37a9f48478a762bd1cfc574bcd56fec` |

All six shipped executables embed Go 1.26.10. Each binary scan completed with no
finding records using govulncheck v1.9.0. The actual compiler's verification,
Darwin-root and GODEBUG-table source hashes match the official Go 1.26.10 tag.
Both Go modules passed vet, unit and race checks; root helper tests passed.
Twenty-nine focused fixtures passed with zero skips under PHP/Node UID 1000,
including the four synthetic manifest signatures. The separately retained
`c9247e42` PR build has its own source identity; its four Linux executable bytes
match the shipping set. It is not relabeled as the deployed-source set.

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

## Existing publication path and release gates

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
tokens, values or key metadata were exported by that inspection. The ordinary
Linux block uses literal `array(...)`; the Mac block uses `[...]`. The ordinary
setter now accepts both spellings without changing the existing missing-block
behavior. A comment/whitespace fixture exercises the array token boundary.

The existing publication sequence remains Linux prepare/validate/publish, followed
by Mac prepare/validate/publish against the now-current Linux config. Each existing
publisher renames both platform artifacts before its one final config rename;
that config commit now changes ordinary and native pins together. Preparing both
stages against the old config would correctly make the second stage stale. The
final four-target state must be independently read back. The mutex change opens
the existing canonical regular file read-only, verifies that the descriptor and
path name the same observed object, takes nonblocking `flock`, and releases the
descriptor without unlinking the file. This replaces the obsolete directory-lock
assumption and matches the current receiver. The production preflight verifies
the actual root-owned `0600` object; the generic helper preserves observed metadata
without adding a fixed mode policy. No runtime API, CLI, channel, automatic update,
signature or artifact/config rename ordering is changed.

The existing `tools/native-release/prepare-config.php` does not support the current
release as a normal input: it hardcodes Mac 0.5.0 at lines 21 and 101, hardcodes
pilot membership at lines 90-91, reads the existing private key at line 83, signs
manifests at lines 64/111, and requires the new artifact bytes already published at
line 110. Its whole-config `var_export` at line 119 would freeze included values.
At the base revision the literal pin helper only handled string/boolean leaves
in one named block; it supplied no nested release-tuple/size update operation.
The legacy preparation tool is not invoked by this repair. The existing ordinary
renderers can stage metadata coherently without a publication-time private-key
read or manual signature operation. Focused synthetic tests use temporary fixture
keys to verify the unchanged manifest/open/sign contract. They do not invoke an
endpoint or use production signing authority. The expanded PR is limited to eighteen
explicitly owned files, including its focused tests and this note.

The existing publication scripts unconditionally create immediate rollback copies
of the live config and artifacts in their `backup`/`install` blocks. The batch
accepts existing backup material and excludes new pre-update capture. Existing
accepted recovery matching the five current native targets is unknown; the named
PR 753 app/DB recovery index excludes those five files and proves no native
coverage. No broader backup search was performed. These tools have no reuse input.
The smallest normal-path exception is nine copies totaling 19,545,017 logical
bytes plus two generated receipts totaling 690 bytes, with no Companion copies.
The Mac config recovery copy must be the known post-Linux config, not the original
pre-Linux config. A final packet must bind the frozen flock publishers, affected
fixture proof and current inputs, and obtain the explicit human exception before
any production stage or recovery copy. This repair does not bypass the copy
branches. Their existing rollback
directories and publish receipts describe the prior artifact/config tuple. Any
rollback must respect concurrent unrelated config changes and the shared lock.

Publication also requires normal PR/documentation review, exact-head CI, the
agreed integration and deployment owner/sequence, reconciliation of all intervening
portal changes required by the deployed-SHA gate, and verified rollback material.
The accepted post-publication capture must use the established scoped route.

Go build metadata does not prove Apple signing or notarization status. Cross-built
Mac output is an engineering candidate only; it must not overwrite a signed or
notarized public artifact without the same required signature policy being met.
The qualified candidates preserve the observed current signature form. Any later
change to that form requires its existing signing owner. The existing server
Ed25519 manifest mechanism in
`portal/lib/native_update.php` remains unchanged. Publication did not read keys,
manually sign, generate keys, change rollout flags, or invoke endpoint updates.

Offline inspection of the actual inventory copies adds a narrower signature fact:
the pre-rebuild public amd64 had no `LC_CODE_SIGNATURE`; arm64 had one CodeDirectory with
flags `0x20002` (ad-hoc/linker-signed), identifier `a.out`, 1,638 valid SHA-256 page
hashes and no CMS signature slot. This matches Go's ad-hoc linker format, not a
Developer ID CMS signature. No macOS trust or notarization-service test was run.
The published rebuild preserves that form; its arm64 CodeDirectory has 1,647 valid
SHA-256 page hashes and no CMS slot. Future candidates must be compared with the
actual published structure; historical documentation using different artifact
hashes is not current signature proof.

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

The deployed-source Go artifact set is qualified. Final publisher and literal-array
source at `1d2ff918f86452e796ee116d84d78ed621658804` passed all 21 unique affected
cases: 19 ordinary-user cases under UID 1000 plus two root-owned-lock cases under
UID 0, including refusal of a UID 65534 reader. The ordinary phase's two root-only
skips and the root phase's 15 name-selector skips were resolved across the two
phases; no required case was omitted. The synthetic four-manifest signature
assertion was reached under UID 1000. The seven-second stage ended with exit 0,
its SSH process reaped, canonical descriptor released and zero own containers.

PR [#757](https://github.com/Seckcey/8westit_webapp/pull/757) merged normally as
`79c7ec3f93116493a5b01277a333f318c4a42517`; all seven exact-head/default-branch
checks completed successfully before publication. The scoped human rollback-copy
exception and the release lead's finite EC2 window were then granted. The rebuilt
files and coherent ordinary/native config pins were published and read back on
October 24 as recorded below. This was an artifact/config release: the portal's
protected source marker stayed `caa432e3fc2f798fd028b9af90800ea670c0bded`.
Installed endpoint acceptance is **Not tested**, owned by Frankie.

## Actual publication and recovery — October 24, 2026

The same native worker executed the reviewed stock procedure on `milepost-ec2`
(`ip-172-31-31-195`). Pre-publication checks verified the protected source, old config,
all four old artifact hashes/sizes, the eleven qualified carrier hashes, capacity,
and the existing physical shared mutex. A first SSH transport attempt was rejected
at `set` on line 1 because stdin had CRLF endings; no later command ran. The retained
LF-only preflight completed with exit 0 before any stage or recovery copy.

The final carrier was qualified at `1d2ff918f86452e796ee116d84d78ed621658804`
and merged through PR #757. The shipped artifact source remains `caa432e3`, not the
carrier merge commit. No Go rebuild or vulnerability scan ran during publication.
Actual live four-file hashes and sizes match the table above and therefore bind
all six previously qualified embedded Go 1.26.10 compiler records.

| Actual phase | UTC, October 24 | Native exit | Config SHA-256 after phase |
| --- | --- | ---: | --- |
| Linux publisher | 07:09:24 | 0 | `b3d97fba565efd6ab94474f5fb9525ed103585d3abc16851be3d2860b60a26ef` |
| Mac publisher, fresh stage from the known Linux config | 07:10:01 | 0 | `f8d1dce2020fd2114bc6d43449fde442ac0cedbd01fcb16602fb857469e044f9` |

The starting config was `c2bb4d3f1d7a1465f75ad87213e5bc1c29d72e56f51f1f7a272fffa9703311e2`.
All three config states are 23,380 bytes. Each publisher acquired and released its
own descriptor 8 on `/run/lock/8west-deploy.lock`, without an enclosing second
canonical lock. That object remained device/inode `30:26`, root/root, `0600`, one
link; it was never created, replaced or unlinked.

The explicit human exception authorized nine protected normal recovery copies
(19,545,017 logical bytes) and two generated receipts (324 and 366 bytes), totaling
19,545,707 bytes. Existing matching native recovery remained unknown before this
exception; the old PR 753 index was not relabeled as native coverage. The frozen
historical request packet was preserved, with approval recorded separately.
Actual recovery is retained under `/srv/8west/apps/milepost/deploy-state/backups/`:

- `linux-agent-20261024T070924Z-caa432e3fc2f798fd028b9af90800ea670c0bded`:
  original config, both old Debian packages, stage metadata, and generated receipt.
- `mac-agent-20261024T071001Z-caa432e3fc2f798fd028b9af90800ea670c0bded`:
  known post-Linux config, both old Mac binaries, stage metadata, reviewed Mac
  manifest, and generated receipt. No Companion copy was made.

All nine actual retained members matched the approved hashes and sizes. The final
receipt retains historical packet `recovery.files.provenance` descriptions,
including forecasts; those descriptions are not relabeled as live observations.
Actual nine-file proof is the separate post-publisher hash/size readback and its
recorded successful exits. A future rollback must first admit the current source/config/artifact state under the same
canonical mutex, then restore the matching Mac set before the Linux set, config
last for each platform. Unknown or partial outcomes require inspection before
selecting an inverse; neither publisher was replayed here.

After both publishers exited, a separate read-only descriptor 9 acquired the same
canonical mutex for coherent final readback and capture. The ordinary service UID
1601 loaded the existing runtime bootstrap, checked both ordinary delivery pins
and all four native tuples (exact path, version, size, SHA-256 and source), and
successfully opened all four files through `mp_native_release_open`. The Linux
ordinary source and package version also matched. This readback made no DB/auth,
private-key or manual signature call and did not execute an agent.

The protected post-publication archive is retained at
`/var/backups/milepost-native-go-security-20261023-01a16bbd/post-update.tar.gz`:
10,696,834 bytes, SHA-256
`9c96a7a9ffa6aa854554aeb759797c24933e3742bb74e0aceaf2b9668f12438d`,
root/root `0600` inside a physical root/root `0700` directory. Stock gzip integrity,
exact member-set/type checks and all eleven inner hashes passed with exit 0.
Its twelve regular members are the final config, four artifacts, two qualified
release manifests, two publish receipts, two qualification receipts and
`SHA256SUMS`. No private archive or raw config was downloaded to the desktop.
A separate root-protected `publication-receipt.json` beside the archive binds the
actual evidence without a self-hash cycle: 12,015 bytes, SHA-256
`19c679d9a64ec5223eaf07fe7701dab0553455fbd0a3012d6f041c8d6354dacf`.

Both task-created private stage directories were removed by the reviewed literal
cleanup, and their absence was read back. Normal recovery, post capture, carrier
and input bundles remain retained. The final fresh nonblocking lock probe at
07:10:59 UTC succeeded, unlocked and closed; all SSH commands were reaped. No
Engine resources were used and the finite release claim was released.

Served HTTP downloads are **Not tested**: supported routes require real enrollment,
ticket or agent authorization. No fake enrollment, new share/ticket, secret
extraction or endpoint command was used to manufacture download evidence. Installed
fleet acceptance, macOS trust and notarization are **Not tested**. Existing server
Ed25519 signing is unchanged; no key read or manual signing operation occurred.
Flags, versions, pilot membership and Companion were unchanged. Published files,
runtime readability and installed endpoint acceptance remain separate evidence.
