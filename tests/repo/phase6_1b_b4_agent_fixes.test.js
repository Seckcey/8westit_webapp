'use strict';
/**
 * Phase 6.1b b4 — agent 1.13.0 defect fixes: F1 (KFM known folders), F4 (watcher overflow),
 * F2 (canary coverage + top-up).
 *
 * THE PIN THAT MATTERS MOST — the guard-relocation clause of founder ruling B4-R1(a):
 * per-user known-folder resolution needs registry READS, which the 6.1b sensing-only
 * closed-world guard forbids inside RwCanary.cs. The ruled shape: the resolution lives in a
 * NEW file (KnownFolders.cs) so the existing guard keeps its exact meaning unmodified — and
 * THIS file is the matching closed-world pin over KnownFolders.cs, asserting the SAME
 * forbidden list MINUS /Registry/ and /advapi/i. Those two are the single authorized
 * exception, and ONLY because the access is READ-ONLY (asserted below). Moving canary code
 * to a sibling file must never silently escape the sensing-only doctrine.
 */
const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');
const { REPO_ROOT } = require('./_helpers');

const readN = (rel) => fs.readFileSync(path.join(REPO_ROOT, rel), 'utf8').replace(/\r\n/g, '\n');
const KF = readN('agent/EightWestAgent/KnownFolders.cs');
const RW = readN('agent/EightWestAgent/RwCanary.cs');
const CSPROJ = readN('agent/EightWestAgent/EightWestAgent.csproj');

test('KnownFolders.cs: the same closed world as RwCanary.cs, minus ONLY the ruled registry exception', () => {
  const KFCODE = KF.replace(/\/\/[^\n]*/g, '').replace(/\/\*[\s\S]*?\*\//g, '');
  // The RwCanary forbidden list (phase6_1b_rw_canary.test.js) minus /Registry/ and /advapi/i —
  // the B4-R1(a) exception. Everything else stays forbidden here too: SENSING ONLY.
  for (const forbidden of [/Process\.Start/, /Kill\(/, /INetFw/, /netsh/i, /HttpWebRequest/,
    /WebClient/, /HttpClient/, /DeviceIoControl/, /FSCTL/, /UsnJournal/i, /EventTrace/i]) {
    assert.doesNotMatch(KFCODE, forbidden, `KnownFolders.cs code must not match ${forbidden} — SENSING ONLY`);
  }
  // The exception is READ-ONLY: no write/create/delete registry surface, ever.
  for (const writer of [/\.SetValue\(/, /\.CreateSubKey\(/, /\.DeleteSubKey/, /\.DeleteValue\(/,
    /OpenSubKey\([^)]*,\s*true\)/, /RegistryKeyPermissionCheck\.ReadWriteSubTree/]) {
    assert.doesNotMatch(KFCODE, writer, `KnownFolders.cs must never match ${writer} — registry access is READ-ONLY`);
  }
  // The resolution reads raw values and expands against the TARGET profile (LOCAL SYSTEM trap).
  assert.match(KF, /RegistryValueOptions\.DoNotExpandEnvironmentNames/,
    'User Shell Folders values are read raw — never machine-expanded under LOCAL SYSTEM');
  assert.match(KF, /public static string ExpandAgainstProfile\(string raw, string profilePath\)/,
    'expansion against the target profile is a pure, harness-tested seam');
  // Non-local roots are refused (GPO folder redirection can point at UNC).
  assert.match(KF, /public static bool IsAcceptableLocalRoot\(string path\)/, 'the local-root refusal seam exists');
  assert.match(KF, /StartsWith\(@"\\\\"\)\) return false;/, 'UNC and device-namespace roots are refused');
  // The header must NAME the ruling so a reader knows why this file may touch the registry.
  assert.match(KF, /B4-R1\(a\)/, 'the file header names founder ruling B4-R1(a) — the authorization for the exception');
  // And no OTHER agent file quietly gained registry access to ride this exception.
  assert.ok(!/\bRegistry\b/.test(RW.replace(/\/\/[^\n]*/g, '').replace(/\/\*[\s\S]*?\*\//g, '')),
    'RwCanary.cs stays registry-free — the existing sensing-only guard keeps its exact meaning');
});

test('F1: RwCanary consumes resolved roots — repeatable, volume-true, never literal', () => {
  assert.match(RW, /KnownFolders\.ResolveUserDocumentRoots\(\)/, 'roots come from KnownFolders, per pass (repeatable)');
  assert.match(RW, /public static Dictionary<string, List<string>> BucketRootsByVolume\(/,
    'roots bucket by the RESOLVED volume (the metric instance must never lie about the volume)');
  assert.doesNotMatch(RW, /Path\.Combine\(volumeRoot, "Users"\)/, 'the literal \\Users\\<user> path-building is GONE (the F1 defect)');
  assert.doesNotMatch(RW, /DriveInfo\.GetDrives/, 'volumes derive from resolved roots + persisted state, not a drive walk');
});

test('F4: the watcher can no longer go silently deaf', () => {
  assert.match(RW, /InternalBufferSize = 65536/, '64 KB buffer (the documented practical maximum benefit)');
  assert.match(RW, /w\.Error \+= \(s, e\) => Interlocked\.Increment\(ref vs\.OverflowCount\);/,
    'overflow is COUNTED, never swallowed');
  assert.match(RW, /public static List<KeyValuePair<string, double>> AssembleVolumeSamples\(/,
    'the honesty rules live in one pure, harness-pinned seam');
  const seam = RW.slice(RW.indexOf('AssembleVolumeSamples('));
  assert.ok(seam.indexOf('if (overflowCount > 0)') >= 0 && seam.indexOf('"rw_watch_overflow"') >= 0,
    'an overflowed window emits rw_watch_overflow INSTEAD of a knowingly-undercounted velocity');
});

test('F2: under-planting is never silent, and a bare volume never fabricates health', () => {
  assert.match(RW, /"rw_canary_count"/, 'the coverage gauge exists');
  assert.match(RW, /if \(canaryCount > 0\)\n\s*list\.Add\(new KeyValuePair<string, double>\("rw_canary_tripped"/,
    'zero canaries => rw_canary_tripped is OMITTED (honest blank), never a fabricated healthy 0');
  assert.match(RW, /if \(vs\.Latch == LatchState\.None\) PlantMissing\(vs, roots, deviceSeed\);/,
    'top-up runs every pass but NEVER while a latch is open (a mid-incident plant could mask it)');
});

test('F5 (b4.1): profile selection is EXCLUSION-based, so Entra ID accounts are never skipped', () => {
  // The dogfood defect: allow-listing S-1-5-21 silently skipped the operator's own Entra ID
  // (S-1-12-1…) profile — the M365 default, i.e. exactly the machines F1 exists to protect.
  assert.match(KF, /public static bool IsRealUserProfileSid\(string sid\)/, 'the profile-selection seam is pure and harness-tested');
  assert.match(KF, /public static bool IsServiceProfilePath\(string profilePath, string windowsDir\)/, 'the service-profile refusal is a pure seam too');
  assert.doesNotMatch(KF.replace(/\/\/[^\n]*/g, '').replace(/\/\*[\s\S]*?\*\//g, ''),
    /StartsWith\("S-1-5-21"/, 'the S-1-5-21 ALLOW-LIST must never come back — it is the F5 defect');
  assert.match(KF, /sid == "S-1-5-18" \|\| sid == "S-1-5-19" \|\| sid == "S-1-5-20"/,
    'refusal is by naming the service SIDs, so any real-user SID form is accepted');
  assert.match(KF, /\.bak/, 'stale .bak ProfileList keys are refused');
  assert.match(RW, /KnownFolders\.ResolveUserDocumentRoots\(\)/, 'RwCanary still consumes the resolver (unchanged)');
});

test('F9 (b4.2): a canary slot falls back to a working root instead of starving', () => {
  // Dogfood defect: a OneDrive KFM Documents folder existed, was not a link, and granted SYSTEM
  // FullControl, yet refused every create. Index-bound placement meant the three slots assigned to
  // it retried it forever and coverage was pinned at 2 of 5 while the sibling Desktop root worked.
  assert.match(RW, /public static List<string> PlantRootOrder\(List<string> roots, int planIndex\)/,
    'the root-preference order is a pure, harness-tested seam');
  assert.match(RW, /foreach \(var dir in PlantRootOrder\(roots, planIndex\)\)/,
    'the single-canary plant walks EVERY root, assigned one first');
  assert.doesNotMatch(RW, /string dir = roots\[i % roots\.Count\];/,
    'index-bound placement with no fallback must never come back — it is the F9 defect');
  assert.match(RW, /private static void ReportShortfall\(VolumeState vs, int failed, int planned\)/,
    'a shortfall is stated in the local log, not merely implied by the coverage metric');
  assert.ok(!/Log\.(Warn|Info)\([^)]*c\.Path/.test(RW) && !/Log\.(Warn|Info)\([^)]*path/.test(RW),
    'no log line may carry a canary path — volume and counts only');
});

test('the version pin moved with the release', () => {
  assert.match(CSPROJ, /<Version>1\.15\.0<\/Version>/, 'agent 1.15.0 (1.13.0 b4 -> 1.13.1 b4.1 F5 -> 1.13.2 b4.2 F9 -> 1.14.0 F6 -> 1.15.0 6.2b, each moved deliberately)');
});
