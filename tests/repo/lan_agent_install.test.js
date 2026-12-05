'use strict';
/**
 * Installing the Milepost agent over the network (lan_deploy) uses only the SIGNED, UNMODIFIED MSI.
 *
 * CLAUDE.md rule 6: a signed MSI is never byte-patched; the enrollment key goes in through
 * msiexec ENROLLKEY=<key>, and the raw key never appears in a URL, a generated .cmd, HTML/JS or
 * logs. These guards keep the retired byte-patching path from coming back and pin the agent's
 * own checks (manifest-only delivery, SHA-256, compiled-in signer pin, no file carrying the key).
 */
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const ROOT = path.resolve(__dirname, '..', '..');
const read = (rel) => fs.readFileSync(path.join(ROOT, rel), 'utf8').replace(/\r\n/g, '\n');

const LIB = read('portal/lib/lan_deploy.php');
const NETWORK = read('portal/public/network.php');
const CAPS = read('portal/lib/capabilities.php');
const AGENT = read('agent/EightWestAgent/LanDeployer.cs');
const WORKER = read('agent/EightWestAgent/Worker.cs');

function walk(dir, out) {
  for (const entry of fs.readdirSync(dir, { withFileTypes: true })) {
    const full = path.join(dir, entry.name);
    if (entry.isDirectory()) walk(full, out);
    else if (/\.(php|js|mjs)$/.test(entry.name)) out.push(full);
  }
  return out;
}

test('the byte-patching installer endpoint is gone and nothing in the portal names it', () => {
  assert.ok(!fs.existsSync(path.join(ROOT, 'portal/public/installer_patched.php')),
    'installer_patched.php byte-patched the enrollment key into the MSI and must not return');
  // portal/tests is excluded: its suite asserts that the file is gone.
  const offenders = walk(path.join(ROOT, 'portal'), [])
    .filter((f) => !path.relative(ROOT, f).split(path.sep).join('/').startsWith('portal/tests/'))
    .filter((f) => fs.readFileSync(f, 'utf8').includes('installer_patched'))
    .map((f) => path.relative(ROOT, f));
  assert.deepEqual(offenders, [], 'no portal file may reference installer_patched');
});

test('queueing an install never reads the key, patches bytes or hashes a template', () => {
  const start = NETWORK.indexOf('function lan_deploy_queue(');
  const body = NETWORK.slice(start, NETWORK.indexOf('\n}\n', start));
  assert.ok(start > 0, 'lan_deploy_queue() must exist');
  for (const forbidden of ['key_value', 'substr_replace', 'agent-template-', 'hash_file', 'ld_placeholder']) {
    assert.ok(!body.includes(forbidden), `lan_deploy_queue() must not use ${forbidden}`);
  }
  assert.match(body, /ld_delivery_not_ready\(cfg\('installer_delivery'\)/, 'the queue refuses unless signed delivery is ready');
  assert.match(body, /ld_manifest_url\(\$baseUrl\)/, 'the job points at the install manifest');
  assert.match(body, /lan_wol_sender_for\(db\(\), \$clientId, \$targets\[0\], \$tenantId, 'lan_deploy'\)/,
    'the sender is chosen inside the acting tenant and required client for the lan_deploy contract');
  assert.ok(!/function ld_placeholder/.test(LIB), 'the enrollment-key placeholder helper must not return to lan_deploy.php');
  const buildAt = LIB.indexOf('function ld_build_payload(');
  const build = LIB.slice(buildAt, LIB.indexOf('\n}\n', buildAt));
  assert.ok(!/'msi_url'|'sha256'|'msi_ticket'|key_value/.test(build), 'the job payload carries no installer URL, hash or key');
});

test('lan_deploy jobs go only to agents that advertise the signed network install', () => {
  assert.match(CAPS, /'lan_deploy'\s+=> \['platforms' => \['windows'\], 'capability' => 'lan_agent_install'\]/,
    'lan_deploy must require lan_agent_install, never lan_scan');
  assert.match(CAPS, /'lan_agent_install'\s+=> \['label' => /, 'the capability is in the registry');
  assert.match(WORKER, /"lan_agent_install",/, 'the Windows agent advertises it');
});

test('the agent installs only the manifest-named, size/hash-checked, pin-signed MSI', () => {
  assert.match(AGENT, /public const string PinnedPublisherName = "8 West Ventures, LLC";/);
  assert.match(AGENT, /public const string ManifestPath = "\/installer_manifest\.php";/);
  assert.match(AGENT, /public const string ArtifactPath = "\/installer_artifact\.php";/);
  const verified = AGENT.slice(AGENT.indexOf('private static bool InstallerVerified('),
    AGENT.indexOf('private static bool SignatureMatchesPin('));
  assert.match(verified, /installer\.Length != m\.Bytes/, 'size checked on the held handle against the manifest');
  assert.match(verified, /actual != m\.Sha256/, 'SHA-256 checked against the manifest');
  assert.match(verified, /SignatureMatchesPin\(installer, out error\)/, 'signer pin checked while the source handle stays open and its refusal reason is preserved');
  const pin = AGENT.slice(AGENT.indexOf('private static bool SignatureMatchesPin('), AGENT.indexOf('private static bool WinTrustValid('));
  assert.match(pin, /typeof\(LanDeployer\)\.Assembly\.Location/, 'the pin is the certificate that signed this agent');
  assert.match(pin, /SignerMatchesPin\(/);
  assert.ok(!/authenticode|allowed_thumbprints|expected_publisher/i.test(
    AGENT.slice(AGENT.indexOf('public static bool TryParseManifest('), AGENT.indexOf('public static bool SignerMatchesPin('))),
    "the manifest's own signing policy is never trusted by the agent");
  assert.match(AGENT, /req\.AllowAutoRedirect = false;/, 'ticket requests never follow redirects');
});

test('no file on the target or in the agent carries the enrollment key', () => {
  assert.ok(!/RemoteCmd/.test(AGENT), 'the .cmd wrapper must not return');
  assert.ok(!/File\.WriteAllText\(/.test(AGENT), 'the deployer writes no text files at all');
  assert.ok(!/\.cmd"/.test(AGENT), 'no .cmd file name may appear');
  assert.match(AGENT, /new ManagementPath\("Win32_Product"\)/, 'the only install path is Win32_Product.Install');
  assert.ok(!/Win32_Process|msiexec\.exe|cmd\.exe|ERRORLEVEL/.test(AGENT),
    'no command-line install path may exist: the key must never be on a command line');
  assert.match(AGENT, /inParams\["Options"\] = properties;/, 'the key travels as a method argument');
  // The key never reaches a log line, an output line or an error string.
  for (const line of AGENT.split('\n').filter((l) => /Log\.(Info|Warn|Error)\(|new TargetOutcome\(|error = /.test(l))) {
    assert.ok(!/EnrollmentKey|properties|mKey/.test(line), `a log/output/error line must not carry the key: ${line.trim()}`);
  }
});

test('a refused password is never tried again on another computer in the same job', () => {
  assert.match(AGENT, /public bool StoredRejected;/);
  assert.match(AGENT, /public bool PromptRejected;/);
  assert.match(AGENT, /prompt\.State = RejectAuth\(prompt\.State, mode\)/,
    'production uses the same pure job-wide transition as the agent harness');
  assert.match(AGENT, /hasStoredCreds && !state\.StoredRejected/);
  assert.match(AGENT, /!state\.PromptRejected && !state\.PromptCancelled/);
  assert.match(AGENT, /case 86:/);
  assert.match(AGENT, /case 2202:/);
});

test('verified installer bytes stay protected through every target copy', () => {
  assert.match(AGENT, /ProtectedRuntimeStaging\.CreateFilePath\("lan-deploy", "\.msi"\)/);
  assert.match(AGENT, /ProtectedRuntimeStaging\.TryValidateLaunchPathForExecution\(msiPath/);
  assert.match(AGENT, /new FileStream\(path, FileMode\.Open, FileAccess\.Read, FileShare\.Read\)/);
  assert.match(AGENT, /Sha256Of\(installer\)/);
  assert.match(AGENT, /WinTrustValid\(installer\.Name, installer\.SafeFileHandle\.DangerousGetHandle\(\), out var trustError\)/);
  assert.match(AGENT, /CopyInstaller\(installer, destination\)/);
  assert.ok(!/File\.Copy\(|File\.Move\(/.test(AGENT), 'the verified source is never reopened or moved for a copy');
});

test('target staging is created atomically with its protected ACL and never adopts an existing folder', () => {
  assert.match(AGENT, /Guid\.NewGuid\(\)\.ToString\("N"\)/);
  assert.match(AGENT, /O:BAG:BAD:P\(A;OICI;FA;;;SY\)\(A;OICI;FA;;;BA\)/);
  assert.match(AGENT, /CreateDirectoryW\(path, ref security\)/);
  assert.match(AGENT, /RequireNewTargetDirectory\(CreateTargetDirectory\(staging\.Directory\)\)/);
  assert.match(AGENT, /if \(createError != 0\) throw new Win32Exception\(createError\)/);
  assert.match(AGENT, /new FileStream\(staging\.Msi, FileMode\.CreateNew/);
  assert.match(AGENT, /if \(directoryCreated && !TryCleanupTargetStaging\(staging\.Directory, staging\.Msi, msiCreated, markerCreated\)\)/);
  assert.match(AGENT, /if \(msiCreated\) File\.Delete\(msi\);\s+if \(markerCreated\) File\.Delete\(Path\.Combine\(directory, LanDeployStaging\.MarkerName\)\);\s+Directory\.Delete\(directory, recursive: false\)/);
});

test('revocation refusal and the prompt handle list are wired into the production boundaries', () => {
  assert.match(AGENT, /Revocation = 1,[\s\S]*?Flags = 0x80/, 'the whole-chain revocation policy is unchanged');
  assert.match(AGENT, /return SignatureTrustAccepted\(WinVerifyTrust\(/, 'the tested status decision controls the real trust check');
  assert.match(AGENT, /new LanDeployPromptHandles\(hInput, hWrite\)/);
  assert.match(AGENT, /si\.StartupInfo\.cb = Marshal\.SizeOf\(typeof\(STARTUPINFOEX\)\)/);
  assert.match(AGENT, /si\.lpAttributeList = inherited\.AttributeList/);
  assert.match(AGENT, /true, CREATE_NO_WINDOW \| EXTENDED_STARTUPINFO_PRESENT/);
  assert.match(AGENT, /finally\s*\{\s*inherited\?\.Dispose\(\)/);
  assert.ok(!AGENT.includes('GetStdHandle('), 'service standard handles are not borrowed for the child');
});

test('best-effort reclaim cannot pin system folders across the target copy or install', () => {
  const attempt = AGENT.slice(AGENT.indexOf('private static TargetOutcome AttemptInstall('),
    AGENT.indexOf('public static bool TryCleanupTargetStaging('));
  assert.match(attempt, /LanDeployStaging\.ReclaimOld\(staging\.Root, true, DateTime\.UtcNow, Log\.Info\);/);
  assert.ok(!/PinDirectories|stagingRootPins/.test(attempt), 'only the short-lived reclaim and marker operations own pins');
  assert.ok(attempt.indexOf('ReclaimOld(') < attempt.indexOf('CreateTargetDirectory('));
  assert.ok(attempt.indexOf('MarkCreated(') < attempt.indexOf('CopyInstaller('));
});

test('the credential reader is never inheritable and only child ends are enabled immediately before launch', () => {
  const prompt = AGENT.slice(AGENT.indexOf('private static bool TryPromptForCreds('),
    AGENT.indexOf('private static string DrainPipe('));
  assert.match(prompt, /LanDeployPromptHandles\.CreatePipe\(out hRead, out hWrite\);/);
  assert.match(prompt, /LanDeployPromptHandles\.CreatePipe\(out hInput, out hInputWrite\);/);
  assert.ok(!/bInheritHandle\s*=\s*true|SetHandleInformation/.test(prompt), 'the parent never enables its own pipe ends');
  assert.match(prompt, /inherited\.EnableInheritance\(\);[^\n]*\n\s*if \(!CreateProcessAsUser/);
  assert.match(prompt, /CloseHandle\(hWrite\); hWrite = IntPtr\.Zero;\s+CloseHandle\(hInput\); hInput = IntPtr\.Zero;/,
    'the parent closes both inheritable child ends immediately after launch');
});

test('WMI resolves the package under the target Windows directory through the install scope', () => {
  const wmi = AGENT.slice(AGENT.indexOf('private static WmiResult WmiProductInstall('),
    AGENT.indexOf('/* ================= one-time interactive credential prompt'));
  assert.match(wmi, /var scope = ConnectScope\(staging\.Ip, useCreds, user, pass\);/);
  assert.match(wmi, /new ManagementObject\(scope, new ManagementPath\("Win32_OperatingSystem=@"\)/);
  assert.match(wmi, /os\.Get\(\);\s+packagePath = staging\.PackageLocation\(os\["WindowsDirectory"\] as string\);/);
  assert.match(wmi, /new ManagementClass\(scope, new ManagementPath\("Win32_Product"\)/);
  assert.match(wmi, /inParams\["PackageLocation"\] = packagePath;/);
  assert.ok(wmi.indexOf('os.Get();') < wmi.indexOf('cls.InvokeMethod('), 'resolve the OS directory before invoking Install');
  const paths = AGENT.slice(AGENT.indexOf('public sealed class TargetStagingPaths'), AGENT.indexOf('public static DirectorySecurity TargetStagingAcl'));
  assert.ok(!/C:\\Windows|Environment\./.test(paths), 'no guessed drive or sender environment may supply the target path');
});

test('failed staging cleanup reaches the target result without relaxing the ACL', () => {
  assert.match(AGENT, /if \(outcome != null\) outcome\.StagedFolderLeft = true;/);
  assert.match(AGENT, /stagedFolderLeft \|= res\.StagedFolderLeft;\s+res\.StagedFolderLeft = stagedFolderLeft;/,
    'an auth retry must retain a preceding attempt\'s cleanup warning');
  assert.match(AGENT, /StagedFolderLeft = stagedFolderLeft/);
  assert.match(AGENT, /public string ResultDetail => Detail \+ \(StagedFolderLeft \? "; staged folder left" : ""\);/);
  assert.match(AGENT, /\.Append\(o\.ResultDetail\)/);
  const cleanupAt = AGENT.indexOf('public static bool TryCleanupTargetStaging(');
  const cleanup = AGENT.slice(cleanupAt, AGENT.indexOf('\n        // CreateDirectoryW', cleanupAt));
  assert.ok(!/SetAccessControl|SetAccessRuleProtection|TargetStagingAcl/.test(cleanup), 'cleanup must never change permissions');
  assert.ok(!/ex\.Message|ex\.ToString/.test(cleanup), 'cleanup must never expose exception details');
});

test('the sender checks its own /24 before any TCP, SMB or WMI target access', () => {
  const deploy = AGENT.slice(AGENT.indexOf('private static TargetOutcome DeployToTarget('),
    AGENT.indexOf('private static TargetOutcome AttemptInstall('));
  assert.match(deploy, /TryNormalizeTarget\(ip, out var normalized\)/);
  assert.ok(deploy.indexOf('IsOnSenderSubnet(') < deploy.indexOf('TcpOpen('));
  assert.match(AGENT, /var staging = new TargetStagingPaths\(ip\);\s+ip = staging\.Ip;/);
  assert.ok(!/LanScanner\.IsIpv4\(/.test(AGENT), 'permissive IP parsing must not reach target paths');
});

const installDir = 'agent/EightWestAgent/LanInstall';
const newInstallFiles = [
  'IRemoteStarter.cs', 'RemoteTaskStarter.cs', 'LanInstallStaging.cs', 'LanInstaller.cs', 'LanInstallProgress.cs',
];

function sourceFiles(dir) {
  return fs.readdirSync(path.join(ROOT, dir), { withFileTypes: true }).flatMap(entry => {
    const file = path.posix.join(dir, entry.name);
    if (entry.isDirectory()) return ['.git', 'node_modules', 'bin', 'obj'].includes(entry.name) ? [] : sourceFiles(file);
    return entry.isFile() ? [file] : [];
  });
}

test('G1 LAN install uses no WMI, interactive prompt, shell or generated command files', () => {
  for (const file of sourceFiles(installDir)) {
    assert.doesNotMatch(read(file), /System\.Management|Win32_|credprompt|ManagementScope|ENROLLKEY|Process\.Start|\.cmd"|File\.WriteAllText\(/i, file);
  }
});

test('G2 LAN install diagnostics and release code have no secret or test-hook escape hatch', () => {
  for (const name of newInstallFiles) {
    const code = read(installDir + '/' + name);
    assert.doesNotMatch(code, /\.Message\b|\bex\.ToString\s*\(|Environment\.GetEnvironmentVariable|#if|ForTests/, name);
    for (const line of code.split('\n').filter(line => /\bLog\./.test(line))) {
      assert.doesNotMatch(line, /arguments|xml|pass|token|user/i, name);
    }
  }
});

test('G3 the v2 polling branch sends its result through the durable outbox', () => {
  assert.match(WORKER, /"lan_agent_install",\s*"lan_agent_install_v2",/);
  const start = WORKER.indexOf('if (type == "lan_install")');
  const end = WORKER.indexOf('continue;', start);
  assert.ok(start > WORKER.indexOf('if (type == "lan_deploy")') && end > start);
  const branch = WORKER.slice(start, end);
  assert.match(branch, /LanInstaller\.Run\(/);
  assert.match(branch, /CompletePolledJob\([^;]*"lan_install"\)/);
  assert.doesNotMatch(branch, /new ApiClient\(|\.Message/);
});

test('G4 task expiry, restricted DACL, create-only registration and offline revocation source', () => {
  const code = read(installDir + '/RemoteTaskStarter.cs');
  for (const value of ['D:P(A;;FA;;;SY)(A;;FA;;;BA)', '2000-01-01T00:00:00Z', 'PT0S']) {
    assert.ok(code.includes('"' + value + '"'), value);
  }
  assert.match(code, /const int CreateOnly = 2;/);
  assert.doesNotMatch(code, /,\s*6\s*,/);
  // Both direct and late-bound calls must use TASK_CREATE for their third argument.
  const registrations = [...code.matchAll(/(?:\bRegisterTask\s*\(|"RegisterTask"\s*,)([^;]*)/g)];
  if (!registrations.length) assert.match(code, /public RemoteSession Connect\([^)]*\)\s*=>\s*throw new NotImplementedException\(\);/,
    'a starter with a completed Connect must have a create-only registration');
  for (const [, args] of registrations) assert.match(args, /^\s*[^,]+,\s*[^,]+,\s*(?:2|CreateOnly)\s*,/);
  const owners = sourceFiles('agent/EightWestAgent').filter(file => file.endsWith('.cs')
    && read(file).includes('"package_revocation_offline"')).sort();
  assert.deepEqual(owners, [installDir + '/IRemoteStarter.cs', installDir + '/LanInstallPackage.cs']);
});

test('G5 verified Fetch is the sole release entry to RunTargets', () => {
  const code = read(installDir + '/LanInstaller.cs').replace(/\/\*[\s\S]*?\*\/|\/\/[^\n]*/g, '');
  const fetches = [...code.matchAll(/\bLanInstallPackage\.Fetch\s*\(/g)];
  assert.equal(fetches.length, 1, 'Run must fetch and verify the package once');
  const declaration = /\b(?:internal|private)\s+static\s+List<TargetResult>\s+RunTargets\s*\(/g;
  assert.equal([...code.matchAll(declaration)].length, 1);
  const calls = [...code.replace(declaration, match => ' '.repeat(match.length)).matchAll(/\bRunTargets\s*\(/g)];
  assert.equal(calls.length, 1, 'one call in the release runner');
  assert.ok(calls[0].index > fetches[0].index, 'the verified fetch precedes the call');
  for (const file of sourceFiles('agent/EightWestAgent').filter(f => f.endsWith('.cs') && f !== installDir + '/LanInstaller.cs')) {
    assert.doesNotMatch(read(file), /\bLanInstaller\.RunTargets\s*\(/, file);
  }
});

test('G5 the required target budget starts at the clock read before the verified fetch', () => {
  const source = read(installDir + '/LanInstaller.cs').replace(/\/\*[\s\S]*?\*\/|\/\/[^\n]*/g, '');
  const run = source.match(/\binternal static JobResult Run\([^)]*\)\s*\{([\s\S]*?)\n        \}/)?.[1];
  assert.ok(run, 'locate the release Run method');
  assert.match(source, /\bRunTargets\([^)]*,\s*DateTime\s+\w+\s*\)/, 'the caller must supply a non-null job start');
  const clock = /\b(?:DateTime|var)\s+(\w+)\s*=\s*DateTime\.UtcNow\s*;/.exec(run);
  const fetch = run.indexOf('LanInstallPackage.Fetch(');
  const dispatch = /\bRunTargets\s*\(([^()]*)\)/.exec(run);
  assert.ok(clock && dispatch && clock.index < fetch && fetch < dispatch.index, 'start clock, verify download, dispatch');
  const args = dispatch[1].split(',').map(arg => arg.trim());
  assert.equal(args.length, 5);
  assert.equal(args[4], clock[1], 'dispatch receives the captured timestamp');
  const intervening = run.slice(clock.index + clock[0].length, dispatch.index);
  assert.doesNotMatch(intervening, new RegExp('\\b' + clock[1] + '\\s*[+\\-]?=(?!=)|\\b(?:ref|out)\\s+' + clock[1] + '\\b'));
});

test('G6 the assertion harness is absent from shipped installers and WiX components', () => {
  const files = sourceFiles('agent/installer').filter(file => !file.startsWith('agent/installer/tests/')
    || file.endsWith('.wxs'));
  for (const file of files) assert.doesNotMatch(read(file), /EightWestAgent\.Tests/i, file);
  for (const file of sourceFiles('.').filter(file => file.endsWith('.wxs') && !files.includes(file))) {
    const xml = read(file).replace(/<!--[\s\S]*?-->/g, '');
    for (const [component] of xml.matchAll(/<Component\b[^>]*(?:\/>|>[\s\S]*?<\/Component>)/g)) {
      assert.doesNotMatch(component, /EightWestAgent\.Tests/i, file);
    }
  }
});
